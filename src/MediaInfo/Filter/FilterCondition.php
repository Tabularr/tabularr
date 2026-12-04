<?php

declare(strict_types=1);

namespace App\MediaInfo\Filter;

use App\Core\Utils\Cast;
use App\Core\Utils\LanguageMatcher;

/**
 * One `mediainfo:` condition of a run's filter, such as `Audio[2].Language=en`, as the
 * per-file check and the SQL prefilter both read it.
 *
 * The two readers share this parse, the preset expansion and {@see passes()}, so the
 * prefilter and the check cannot read one condition two ways. A Language key's equality
 * and inequality tests match by language through {@see LanguageMatcher}, as the tasks do.
 */
final readonly class FilterCondition
{
    /** The operators in the order a tie at one position resolves, longest spelling first. */
    public const array OPERATORS = ['!==', '==', '>=', '<=', '!=', '!~', '>', '<', '=', '~'];

    /** The operators a Language key tests by language rather than as text. */
    public const array LANGUAGE_OPERATORS = ['=', '==', '!=', '!=='];

    /** The track types a condition can name. Any other leading word names a General key. */
    public const array TRACK_TYPES = ['General', 'Video', 'Audio', 'Text', 'Menu', 'Chapters', 'Image', 'Other'];

    /** @var array<string, list<string>> */
    private const array PRESETS = [
        'hevc'          => ['mediainfo:Video.Format=HEVC'],
        'av1'           => ['mediainfo:Video.Format=AV1'],
        'highfps'       => ['mediainfo:General.FrameRate>30'],
        'hdr'           => [
            'mediainfo:Video.Format=HEVC',
            'mediainfo:Video.colour_primaries=BT.2020',
        ],
        'multi_audio'   => ['mediainfo:General.AudioCount>1'],
        'english_audio' => ['mediainfo:Audio[1].Language=en'],
        'no_subs'       => ['mediainfo:Text.Format='],
    ];

    /**
     * @param string|null $problem Why the condition passes no file, or null for a well-formed one.
     * @param int|null $index The 1-based track the condition tests. Null names no track, which
     *                        is how a field the grammar cannot split reads.
     * @param string $expected The value to compare with, already read as a language when
     *                         `$languageKey` holds.
     */
    private function __construct(
        public string  $expression,
        public ?string $problem,
        public string  $trackType = 'General',
        public ?int    $index = null,
        public bool    $wildcard = false,
        public string  $key = '',
        public string  $operator = '=',
        public string  $expected = '',
        public bool    $languageKey = false,
    ) {}

    /** Reads `$expression`, the condition after its `mediainfo:` prefix. */
    public static function parse(string $expression): self
    {
        $operator = null;
        $position = false;
        foreach (self::OPERATORS as $candidate) {
            $found = strpos($expression, $candidate);
            if ($found !== false && ($position === false || $found < $position)) {
                $position = $found;
                $operator = $candidate;
            }
        }
        if ($operator === null) {
            return new self($expression, "Filter has no valid operator: '{$expression}'");
        }

        $position = (int) $position;
        $left = trim(substr($expression, 0, $position));
        $expected = trim(substr($expression, $position + strlen($operator)));
        if ($left === '') {
            return new self($expression, "Malformed filter: '{$expression}'");
        }

        $index = null;
        $trackTypeRaw = '';
        $trackType = 'General';
        $key = $left;
        $wildcard = false;
        if (preg_match('/^([A-Za-z]+)(\[(\*|\d+)\])?(?:\.(.+))?$/', $left, $m)) {
            $trackTypeRaw = $m[1];
            $trackType = ucfirst(strtolower($trackTypeRaw));
            $index = 1;
            if (isset($m[3]) && $m[3] !== '') {
                if ($m[3] === '*') {
                    $wildcard = true;
                } else {
                    $index = (int) $m[3];
                    if ($index < 1) {
                        return new self($expression, "Track index must be >= 1 in '{$expression}'");
                    }
                }
            }
            $key = isset($m[4]) ? trim($m[4]) : $trackTypeRaw;
        }

        // An unrecognized track type is read as a bare key on the General track, which is
        // what an expression like `Duration > 60` means.
        if (!in_array($trackType, self::TRACK_TYPES, true)) {
            $trackType = 'General';
            $key = trim($trackTypeRaw);
        }

        $languageKey = strcasecmp($key, 'Language') === 0;

        return new self(
            expression : $expression,
            problem    : null,
            trackType  : $trackType,
            index      : $index,
            wildcard   : $wildcard,
            key        : $key,
            operator   : $operator,
            expected   : $languageKey ? self::normalizeLanguage($expected) : $expected,
            languageKey: $languageKey,
        );
    }

    /**
     * The run's raw filters as the conditions they resolve to. Each is trimmed, loses a
     * `:print` suffix and has its `preset:` expanded. `printed` maps a condition marked to
     * print, without its prefix, to the field it prints, and `unknownPresets` names each
     * preset no definition matched, which then contributes nothing.
     *
     * @param array<string> $rawFilters
     * @return array{conditions: list<string>, printed: array<string, string>, unknownPresets: list<string>}
     */
    public static function expand(array $rawFilters): array
    {
        $filters = [];
        $printed = [];
        foreach ($rawFilters as $rawFilter) {
            $filter = trim($rawFilter);
            $shouldPrint = false;
            if (preg_match('/^(.*?):print$/i', $filter, $m)) {
                $filter = trim($m[1]);
                $shouldPrint = true;
            }
            if ($filter === '') {
                continue;
            }
            $filters[] = $filter;
            if ($shouldPrint) {
                $condition = substr($filter, 10);
                $field = preg_split('/!==|==|>=|<=|!=|!~|>|<|=|~/', $condition, 2)[0] ?? $condition;
                $printed[$condition] = trim($field);
            }
        }

        $conditions = [];
        $unknownPresets = [];
        foreach ($filters as $filter) {
            if (!str_starts_with($filter, 'preset:')) {
                $conditions[] = $filter;
                continue;
            }
            $name = strtolower(substr($filter, 7));
            $preset = self::PRESETS[$name] ?? null;
            if ($preset === null) {
                $unknownPresets[] = $name;
                continue;
            }
            array_push($conditions, ...$preset);
        }

        return ['conditions' => $conditions, 'printed' => $printed, 'unknownPresets' => $unknownPresets];
    }

    /**
     * Whether the condition tests a language by its meaning: `=`, `==`, `!=` or `!==` on a
     * Language key, which {@see LanguageMatcher} decides. `~` and `!~` test the tag as text.
     */
    public function matchesByLanguage(): bool
    {
        return $this->languageKey && in_array($this->operator, self::LANGUAGE_OPERATORS, true);
    }

    /**
     * The codes a language test selects: the expected value, or `und` for a blank one, so
     * `Language=` keeps an untagged track.
     *
     * @return list<string>
     */
    public function languageSelection(): array
    {
        return [$this->expected === '' ? LanguageMatcher::UNDETERMINED : $this->expected];
    }

    /** Whether the operator passes a value that does not meet its test, as `!=` does. */
    public function negated(): bool
    {
        return in_array($this->operator, ['!=', '!==', '!~'], true);
    }

    /**
     * Whether `$actual`, the value a track holds under the key or blank for no track, passes
     * the condition. A language test asks `$matcher` and passes a list when any value in it
     * matches. Every other test is {@see compare()}, with a language read as
     * {@see normalizeLanguage()} reads it.
     */
    public function passes(mixed $actual, LanguageMatcher $matcher): bool
    {
        if ($this->matchesByLanguage()) {
            $tags = is_array($actual) ? ($actual === [] ? [''] : $actual) : [$actual];
            $matched = false;
            foreach ($tags as $tag) {
                if ($matcher->matches(trim(Cast::toString($tag)), $this->languageSelection())) {
                    $matched = true;
                    break;
                }
            }

            return $this->negated() ? !$matched : $matched;
        }
        if ($this->languageKey) {
            $actual = is_array($actual)
                ? implode(', ', array_map(self::normalizeLanguage(...), $actual))
                : self::normalizeLanguage($actual);
        }

        return self::compare($actual, $this->operator, $this->expected);
    }

    /** A language value as a text test compares it: trimmed, with `und` in any case read as blank. */
    public static function normalizeLanguage(mixed $value): string
    {
        $string = trim(Cast::toString($value));

        return strtolower($string) === 'und' ? '' : $string;
    }

    /**
     * Whether `$actual` meets `$operator` against `$expected`. Two numeric sides compare as
     * numbers. Otherwise `==` and `!==` compare exact strings, `~` and `!~` test for a
     * substring, and every other operator ignores case. An ordering operator never holds
     * for a side that is not a number.
     */
    public static function compare(mixed $actual, string $operator, mixed $expected): bool
    {
        $aStr = is_array($actual) ? implode(', ', array_map(static fn(mixed $v): string => Cast::toString($v), $actual)) : trim(Cast::toString($actual));
        $eStr = is_array($expected) ? implode(', ', array_map(static fn(mixed $v): string => Cast::toString($v), $expected)) : trim(Cast::toString($expected));

        $numericCompare = in_array($operator, ['>', '>=', '<', '<=', '=', '!=', '==', '!=='], true)
            && is_numeric($aStr)
            && is_numeric($eStr);

        if ($numericCompare) {
            $a = (float) $aStr;
            $e = (float) $eStr;
        } elseif ($operator !== '==' && $operator !== '!==') {
            $a = strtolower($aStr);
            $e = strtolower($eStr);
        } else {
            $a = $aStr;
            $e = $eStr;
        }

        return match ($operator) {
            '==', '=' => $a == $e,
            '!==', '!=' => $a != $e,
            '>' => $numericCompare && $a > $e,
            '>=' => $numericCompare && $a >= $e,
            '<' => $numericCompare && $a < $e,
            '<=' => $numericCompare && $a <= $e,
            '~' => str_contains((string) $a, (string) $e),
            '!~' => !str_contains((string) $a, (string) $e),
            default => false,
        };
    }
}

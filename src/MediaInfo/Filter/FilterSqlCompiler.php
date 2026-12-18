<?php

declare(strict_types=1);

namespace App\MediaInfo\Filter;

use App\Core\Database\SharedStrings;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\LanguageMatcher;
use App\MediaInfo\DetailedMediaInfoField;
use App\MediaInfo\MediaInfoDerivation;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Parsing\MediaInfoFieldNames;

/**
 * Compiles a run's MediaInfo filter into a condition on `media_files mf` over the stored
 * MediaInfo tables, so discovery lists only the files that can pass it.
 *
 * The condition keeps every file {@see \App\MediaInfo\Services\FilterEvaluator} passes on the
 * stored rows, and the evaluator still decides each file. A condition on a key no column
 * holds, or a text test of a decimal column, is left to the evaluator, and the rest narrow
 * the files. A live file with no stored MediaInfo is always kept, because the evaluator reads
 * it from disk.
 *
 * Each value test is built as a pair: what may pass and what must pass. They differ only
 * where a text column is compared as a number, because SQL cannot spell PHP's `is_numeric()`.
 * A negated operator swaps the pair, so a negation of a loose test never drops a file.
 */
final class FilterSqlCompiler
{
    /** The characters PHP's `trim()` strips, less NUL, as `RowCast::nullableString()` reads a stored string. */
    private const string TRIMMED = 'char(32, 9, 10, 13, 11)';

    /** @var array<string, string> The table of each track type that has stored rows. */
    private const array TABLES = [
        'General' => 'mediainfo_general_tracks',
        'Video'   => 'mediainfo_video_tracks',
        'Audio'   => 'mediainfo_audio_tracks',
        'Text'    => 'mediainfo_text_tracks',
    ];

    /** @var array<string, class-string> The model each track type's rows hydrate into. */
    private const array MODELS = [
        'General' => MediaInfoGeneral::class,
        'Video'   => MediaInfoVideo::class,
        'Audio'   => MediaInfoAudio::class,
        'Text'    => MediaInfoText::class,
    ];

    /** @var array<string, string> The operator each negated one inverts. */
    private const array NEGATED = ['!=' => '=', '!==' => '==', '!~' => '~'];

    /** @var array<string, array{column: string, kind: string}|null> */
    private array $columns = [];

    public function __construct(
        private readonly LanguageMatcher $languageMatcher,
    ) {}

    /**
     * The prefilter for `$rawFilters`, or null when no condition compiles, so discovery
     * keeps its own source. Placeholders come from `$allocator`.
     *
     * @param array<string> $rawFilters
     */
    public function compile(array $rawFilters, SqlPlaceholderAllocator $allocator): ?FilterPrefilter
    {
        $conditions = FilterCondition::expand($rawFilters)['conditions'];
        $parts = [];
        $compiled = [];
        $perFile = [];
        foreach ($conditions as $filter) {
            $part = $this->term($filter, $allocator);
            if ($part === null) {
                $perFile[] = $filter;
                continue;
            }
            $compiled[] = $filter;
            $parts[] = $part;
        }
        if ($parts === []) {
            return null;
        }

        $condition = SqlFragment::merge(
            '',
            SqlFragment::raw('(NOT EXISTS (SELECT 1 FROM mediainfo_general_tracks unread WHERE unread.media_file_id = mf.id) OR ('),
            SqlFragment::merge(' AND ', ...$parts),
            SqlFragment::raw('))'),
        );

        return new FilterPrefilter($condition, $compiled, $perFile);
    }

    /**
     * What may pass one resolved filter, or null when the evaluator alone can decide it.
     *
     * A condition on a field a fast read can store differently from the detailed read, which
     * {@see DetailedMediaInfoField::forFilterKey()} names, also keeps every file whose stored
     * MediaInfo is a fast read, because the stored value cannot tell such a file out, as a DTS
     * track a fast read did not open may be DTS-HD Master Audio. The run then judges the file by
     * its Detailed MediaInfo, or names it as a file that waits for it.
     *
     * A condition on a value Tabularr works out also keeps every file whose stored value an older
     * version of the rules worked out, because the run works the value out again before it judges
     * the file.
     */
    private function term(string $filter, SqlPlaceholderAllocator $allocator): ?SqlFragment
    {
        $part = $this->storedTerm($filter, $allocator);
        if ($part === null || !str_starts_with($filter, 'mediainfo:')) {
            return $part;
        }
        $condition = FilterCondition::parse(substr($filter, 10));
        if ($condition->problem !== null) {
            return $part;
        }
        $waits = $this->waitsSql($condition);
        if ($waits !== null) {
            $part = self::wrap('(', $part, ' OR ' . $waits . ')');
        }
        if (DetailedMediaInfoField::forFilterKey($condition->trackType, $condition->key) === null) {
            return $part;
        }

        return self::wrap('(', $part, " OR EXISTS (SELECT 1 FROM mediainfo_general_tracks fast WHERE fast.media_file_id = mf.id AND fast.parse_speed = '0'))");
    }

    /**
     * The test that the file waits for the value the condition reads, because its stored value was
     * worked out by an older version of {@see MediaInfoDerivation}'s rules, or null for a value no
     * rule works out. The run works such a file's value out before it judges it, so the stored value
     * cannot tell it out. A language condition also reads the track's language code.
     */
    private function waitsSql(FilterCondition $condition): ?string
    {
        $table = self::TABLES[$condition->trackType] ?? null;
        if ($table === null) {
            return null;
        }
        foreach (MediaInfoFieldNames::forGroup(strtolower($condition->trackType)) as $field => $column) {
            if (strcasecmp($field, $condition->key) !== 0) {
                continue;
            }

            return MediaInfoDerivation::waitsSql($table, $column === 'language' ? 'language_normalized' : $column, 'mf.id');
        }

        return null;
    }

    /** What may pass one resolved filter by the stored values alone, or null when the evaluator alone can decide it. */
    private function storedTerm(string $filter, SqlPlaceholderAllocator $allocator): ?SqlFragment
    {
        // The evaluator passes no file at all for a filter that is not a MediaInfo condition.
        if (!str_starts_with($filter, 'mediainfo:')) {
            return SqlFragment::raw('0');
        }
        $condition = FilterCondition::parse(substr($filter, 10));
        if ($condition->problem !== null) {
            return SqlFragment::raw('0');
        }

        // A file with no track of the type is compared as a blank value.
        $blankPasses = $condition->passes('', $this->languageMatcher);
        $table = self::TABLES[$condition->trackType] ?? null;
        if ($table === null) {
            return SqlFragment::raw($blankPasses ? '1' : '0');
        }
        // The record always holds its one General track, so only the first can be named.
        $general = $condition->trackType === 'General';
        if ($general && !$condition->wildcard && $condition->index !== 1) {
            return SqlFragment::raw('0');
        }
        $column = $this->column($condition->trackType, $condition->key);
        if ($column === null) {
            return null;
        }
        $leaf = $this->leaf($column, $condition, $allocator);
        if ($leaf === null) {
            return null;
        }
        if ($general) {
            return self::wrap("EXISTS (SELECT 1 FROM {$table} t WHERE t.media_file_id = mf.id AND (", $leaf[0], '))');
        }

        if ($condition->wildcard) {
            $tracked = self::wrap("EXISTS (SELECT 1 FROM {$table} t WHERE t.media_file_id = mf.id AND (", $leaf[0], '))');
        } elseif ($condition->index === null) {
            $tracked = SqlFragment::raw('0');
        } else {
            $offset = $allocator->next();
            $tracked = SqlFragment::merge(
                '',
                new SqlFragment(
                    "EXISTS (SELECT 1 FROM {$table} t WHERE t.media_file_id = mf.id"
                    . " AND t.id = (SELECT n.id FROM {$table} n WHERE n.media_file_id = mf.id ORDER BY n.id LIMIT 1 OFFSET {$offset}) AND (",
                    [$offset => [$condition->index - 1, SQLITE3_INTEGER]],
                ),
                $leaf[0],
                SqlFragment::raw('))'),
            );
        }
        if (!$blankPasses) {
            return $tracked;
        }

        return self::wrap("(NOT EXISTS (SELECT 1 FROM {$table} absent WHERE absent.media_file_id = mf.id) OR ", $tracked, ')');
    }

    /**
     * What may and what must pass the condition's value test on track alias `t`, or null
     * when SQL cannot tell. Every fragment is true or false, never NULL, so a negation holds.
     *
     * @param array{column: string, kind: string} $column
     * @return array{0: SqlFragment, 1: SqlFragment}|null
     */
    private function leaf(array $column, FilterCondition $condition, SqlPlaceholderAllocator $allocator): ?array
    {
        $operator = $condition->operator;
        $expected = $condition->expected;
        $sql = $column['column'];

        // A yes-or-no column reads one of three values, so each is tried with the evaluator's own test.
        if ($column['kind'] === 'bool') {
            $states = [];
            foreach (['Yes' => "({$sql} IS NOT NULL AND {$sql} = 1)", 'No' => "({$sql} IS NOT NULL AND {$sql} <> 1)", '' => "{$sql} IS NULL"] as $value => $test) {
                if (FilterCondition::compare($value, $operator, $expected)) {
                    $states[] = $test;
                }
            }
            $fragment = SqlFragment::raw($states === [] ? '0' : '(' . implode(' OR ', $states) . ')');

            return [$fragment, $fragment];
        }

        if ($condition->matchesByLanguage()) {
            return $this->language($column, $condition, $allocator);
        }

        $base = self::NEGATED[$operator] ?? $operator;
        $bounds = $this->positive($column, $base, $expected, $condition->languageKey, $allocator);
        if ($bounds === null || $base === $operator) {
            return $bounds;
        }

        return [self::wrap('NOT (', $bounds[1], ')'), self::wrap('NOT (', $bounds[0], ')')];
    }

    /**
     * A language test as {@see LanguageMatcher::sqlCondition()} builds it over the stored tag
     * and its `language_normalized` twin, or null for a column that has no twin. The tag is
     * trimmed as a stored string reads, and a NULL twin reads as false, so a negation holds.
     *
     * @param array{column: string, kind: string} $column
     * @return array{0: SqlFragment, 1: SqlFragment}|null
     */
    private function language(array $column, FilterCondition $condition, SqlPlaceholderAllocator $allocator): ?array
    {
        if ($column['kind'] !== 'string' || $column['column'] !== 't."language"') {
            return null;
        }
        $tag = "TRIM(COALESCE(t.\"language\", ''), " . self::TRIMMED . ')';
        $matched = self::wrap(
            'COALESCE(',
            $this->languageMatcher->sqlCondition($tag, 't."language_normalized"', $condition->languageSelection(), $allocator),
            ', 0)',
        );
        $fragment = $condition->negated() ? self::wrap('NOT (', $matched, ')') : $matched;

        return [$fragment, $fragment];
    }

    /**
     * The may and must bounds of an operator that is not negated.
     *
     * @param array{column: string, kind: string} $column
     * @return array{0: SqlFragment, 1: SqlFragment}|null
     */
    private function positive(array $column, string $operator, string $expected, bool $languageKey, SqlPlaceholderAllocator $allocator): ?array
    {
        $sql = $column['column'];
        $numeric = is_numeric($expected);
        $comparison = match ($operator) {
            '=', '==' => '=',
            '>', '>=', '<', '<=' => $operator,
            default => null,
        };

        if ($operator === '~' && $expected === '') {
            return self::exact('1');
        }

        if ($column['kind'] === 'string') {
            $text = 'TRIM(COALESCE(CAST(' . $sql . " AS TEXT), ''), " . self::TRIMMED . ')';
            if ($languageKey) {
                $text = "(CASE WHEN LOWER({$text}) = 'und' THEN '' ELSE {$text} END)";
            }
            if ($comparison !== null && $numeric) {
                $value = $allocator->next();
                $test = " AND CAST({$text} AS REAL) {$comparison} CAST({$value} AS REAL))";
                $bindings = [$value => [(float) $expected, SQLITE3_FLOAT]];

                return [
                    new SqlFragment("({$text} GLOB '*[0-9]*'" . $test, $bindings),
                    new SqlFragment("({$text} GLOB '*[0-9]*' AND {$text} NOT GLOB '*[^0-9.]*' AND {$text} NOT GLOB '*.*.*'" . $test, $bindings),
                ];
            }
            if ($comparison !== '=') {
                if ($operator !== '~') {
                    return self::exact('0');
                }
                $value = $allocator->next();

                return self::exact("instr(LOWER({$text}), {$value}) > 0", [$value => [strtolower($expected), SQLITE3_TEXT]]);
            }
            $value = $allocator->next();
            if ($operator === '==') {
                return self::exact("{$text} = {$value}", [$value => [$expected, SQLITE3_TEXT]]);
            }

            return self::exact("LOWER({$text}) = {$value}", [$value => [strtolower($expected), SQLITE3_TEXT]]);
        }

        // An integer or decimal column reads as a number, or as blank when NULL.
        if ($comparison !== null && $numeric) {
            $value = $allocator->next();

            return self::exact("({$sql} IS NOT NULL AND {$sql} {$comparison} CAST({$value} AS REAL))", [$value => [(float) $expected, SQLITE3_FLOAT]]);
        }
        if ($comparison === '=') {
            if ($expected === '') {
                return self::exact("{$sql} IS NULL");
            }

            // No integer reads as a value that is not a number. A decimal's text form is PHP's, which SQL does not spell.
            return $column['kind'] === 'int' ? self::exact('0') : null;
        }
        if ($comparison !== null) {
            return self::exact('0');
        }
        if ($column['kind'] !== 'int') {
            return null;
        }
        $value = $allocator->next();

        return self::exact("instr(COALESCE(CAST({$sql} AS TEXT), ''), {$value}) > 0", [$value => [strtolower($expected), SQLITE3_TEXT]]);
    }

    /**
     * The stored column behind `$key` on the track type, read as the evaluator matches a key,
     * and the type its model property holds. Null for a key no column holds.
     *
     * @return array{column: string, kind: string}|null
     */
    private function column(string $trackType, string $key): ?array
    {
        $cacheKey = $trackType . "\0" . strtolower($key);
        if (array_key_exists($cacheKey, $this->columns)) {
            return $this->columns[$cacheKey];
        }

        $found = null;
        foreach (MediaInfoFieldNames::forGroup(strtolower($trackType)) as $field => $column) {
            if (strcasecmp($field, $key) !== 0) {
                continue;
            }
            $model = self::MODELS[$trackType] ?? null;
            $kind = $model === null ? null : self::kind($model, MediaInfoFieldNames::property($column));
            if ($kind !== null) {
                // A column stored as a shared string id reads the string it names.
                $sharedReference = $column . '_id';
                $found = [
                    'column' => SharedStrings::referenceKind('mediainfo_' . strtolower($trackType) . '_tracks', $sharedReference) === null
                        ? 't."' . $column . '"'
                        : SharedStrings::valueSql('t."' . $sharedReference . '"'),
                    'kind' => $kind,
                ];
            }
            break;
        }

        return $this->columns[$cacheKey] = $found;
    }

    /** @param class-string $model */
    private static function kind(string $model, string $property): ?string
    {
        if (!property_exists($model, $property)) {
            return null;
        }
        $type = (new \ReflectionProperty($model, $property))->getType();
        if (!$type instanceof \ReflectionNamedType) {
            return null;
        }

        return match ($type->getName()) {
            'string' => 'string',
            'int' => 'int',
            'float' => 'float',
            'bool' => 'bool',
            default => null,
        };
    }

    /**
     * @param array<string, array{0: int|float|string|null, 1: int}> $bindings
     * @return array{0: SqlFragment, 1: SqlFragment}
     */
    private static function exact(string $sql, array $bindings = []): array
    {
        $fragment = new SqlFragment($sql, $bindings);

        return [$fragment, $fragment];
    }

    private static function wrap(string $open, SqlFragment $fragment, string $close): SqlFragment
    {
        return SqlFragment::merge('', SqlFragment::raw($open), $fragment, SqlFragment::raw($close));
    }
}

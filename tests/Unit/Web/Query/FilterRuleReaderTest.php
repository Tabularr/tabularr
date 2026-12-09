<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\Cast;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\FilterValueCheck;
use App\MediaTable\Presets\FilterValueChoices;
use App\Web\Presenters\LibraryStatsFilterLinks;
use App\Web\Presenters\LibraryVocabulary;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\FilterRuleReader;
use App\Web\Query\TaskResultColumnSql;
use App\Web\Services\FilterRuleText;
use PHPUnit\Framework\TestCase;

/** What the rule reader takes, the compiler compiles, and what it does not, nothing widens. */
final class FilterRuleReaderTest extends TestCase
{
    /** One value of each kind a field reads, and some no field of a number does. */
    private const array VALUES = [
        'garbage', '5', '1', '0', '4GB', '2Mbps', '1h30m', '2025-01-10', '2025-01', '2025', '7 days ago', '5 years ago', 'linked', 'missing', 'analyzed', 'matched', '1080p', 'SD',
        '@video', 'Alpha', '-1', '1.5', ' ', "it's",
    ];

    /** Every operator some field offers. */
    private const array OPERATORS = [
        'eq', 'neq', 'contains', 'not_contains', 'starts_with', 'ends_with', 'gt', 'gte', 'lt', 'lte', 'is_null', 'is_not_null',
        'has_any', 'has_all', 'has_none', 'has_exactly', 'is_untagged', 'is_tagged', 'contains_token',
    ];

    /**
     * A rule the reader takes compiles to a condition of its own, for every field, operator, and
     * value, and one the compiler cannot compile is none the reader took.
     */
    public function testEveryRuleThatCanBeReadCompiles(): void
    {
        $read = 0;
        $refused = 0;
        foreach (array_keys(MediaTableMetadata::filterFields()) as $key) {
            [$source, $field] = explode('.', $key, 2);
            foreach (self::OPERATORS as $operator) {
                foreach (self::VALUES as $value) {
                    $rule = self::rule($source, $field, $operator, [$value]) + ['resolved_lookup' => ['tag_ids' => [1], 'ids_by_type' => ['radarr' => [1]], 'connection_ids_by_type' => ['radarr' => [1]], 'unresolved' => []]];
                    $applied = FilterRuleReader::read($rule);
                    if (FilterRuleReader::matchesNothing($applied)) {
                        $refused++;
                        continue;
                    }
                    self::assertSame($rule, $applied, "{$key} {$operator} {$value}");
                    $conditions = (new FilterConditionBuilder())->buildFilterConditions([$applied], new SqlPlaceholderAllocator());
                    // A space is text, and no path or format is one.
                    if (trim($value) === '' && !str_starts_with($operator, 'is_')) {
                        continue;
                    }
                    self::assertNotSame([], $conditions, "{$key} {$operator} {$value}");
                    self::assertNotSame('1 = 0', $conditions[0]->sql, "{$key} {$operator} {$value}");
                    $read++;
                }
            }
        }
        self::assertGreaterThan(10_000, $read);
        self::assertGreaterThan(10_000, $refused);
    }

    /**
     * A field that holds a year reads a year counted back from this one, such as `5 years ago`, and a
     * field that holds any other number or a date does not read it as that year.
     */
    public function testARelativeYearIsAValueOfAYearFieldAlone(): void
    {
        $fields = MediaTableMetadata::filterFields();
        foreach (['title.release_year', 'mediamanager_title.year', 'plex_title.year', 'themoviedb_title.year'] as $key) {
            [$source, $field] = explode('.', $key, 2);
            self::assertTrue(($fields[$key]['year'] ?? false) === true, $key . ' holds a year.');
            foreach (['this year', 'last year', '5 years ago', '2020'] as $value) {
                self::assertNull(FilterValueCheck::valueProblem($source, $field, $value, $fields[$key]), $key . ' ' . $value);
            }
            self::assertSame('“5 days ago” is not a number', FilterValueCheck::valueProblem($source, $field, '5 days ago', $fields[$key]));
        }
        self::assertSame('“5 years ago” is not a number', FilterValueCheck::valueProblem('video', 'width', '5 years ago', $fields['video.width']));
        self::assertFalse(isset($fields['video.width']['year']));
    }

    /** A rule that was read is the rule that was written, so its SQL and its key set are what they were. */
    public function testAReadableRuleIsUnchanged(): void
    {
        foreach ([
            self::rule('file', 'file_size', 'gt', ['4GB', 'garbage']),
            self::rule('file', 'file_mtime', 'eq', ['2025[Europe/Paris]', '7 days ago[Europe/Paris]']),
            self::rule('file', 'library_id', 'neq', ['99']),
            self::rule('mediamanager_title', 'tags', 'neq', ['no such tag']),
            self::rule('title', 'title_tags', 'has_none', ['no-such-key']),
            ['track' => 'last'] + self::rule('audio', 'format', 'eq', ['AAC']),
            ['track' => 2] + self::rule('file', 'filename', 'eq', ['x']),
            ['track' => null] + self::rule('audio', 'format', 'eq', ['AAC']),
            self::rule('text', 'service_kind', 'contains_token', ['HI']),
            ['compare_to' => ['source' => 'nope', 'field' => 'nope']] + self::rule('file', 'file_size', 'eq', []),
        ] as $rule) {
            self::assertSame($rule, FilterRuleReader::read($rule, null, new FilterValueChoices(static fn(): array => [], ['movies' => 1])));
        }
    }

    /** A rule with no value matches nothing on every field and operator that takes one, and compiles to it. */
    public function testARuleWithNoValueMatchesNothing(): void
    {
        $checked = 0;
        foreach (MediaTableMetadata::filterFields() as $key => $meta) {
            [$source, $field] = explode('.', (string) $key, 2);
            foreach (array_unique(Cast::toStringList($meta['operators'] ?? [])) as $operator) {
                foreach ([[], ['']] as $values) {
                    $rule = self::rule($source, $field, $operator, $values) + ['resolved_lookup' => ['tag_ids' => [], 'ids_by_type' => [], 'connection_ids_by_type' => [], 'unresolved' => []]];
                    $read = FilterRuleReader::read($rule);
                    if (in_array($operator, FilterValueCheck::VALUELESS_OPERATORS, true)) {
                        self::assertSame($rule, $read);
                        continue;
                    }
                    self::assertSame(FilterValueCheck::NO_VALUE, $read[FilterRuleReader::REASON] ?? null, "{$key} {$operator}");
                    $mkv = ['connector' => 'or'] + self::rule('file', 'file_extension', 'eq', ['mkv']);
                    self::assertStringContainsString('(1 = 0)', (new FilterConditionBuilder())->buildFilterConditions([$mkv, $read], new SqlPlaceholderAllocator())[0]->sql);
                    $checked++;
                }
            }
        }
        self::assertGreaterThan(5_000, $checked);
        self::assertSame('File Size >', FilterRuleText::describe(FilterRuleReader::read(self::rule('file', 'file_size', 'gt', [])), new LibraryVocabulary(true)));
    }

    /** Every list operator keeps what it can read, and a negative one reads all of its list or nothing. */
    public function testAListIsReadInPartWhereThatFindsNoMoreFiles(): void
    {
        $choices = new FilterValueChoices(static fn(): array => ['video' => ['mkv']], ['movies' => 1]);
        $read = static fn(string $source, string $field, string $operator, string ...$values): array => FilterRuleReader::read(
            self::rule($source, $field, $operator, array_values($values)),
            null,
            $choices,
        );

        self::assertSame(['5'], $read('file', 'file_size', 'eq', 'garbage', '5')['values']);
        self::assertSame('“garbage” is not a size', $read('file', 'file_size', 'eq', 'garbage', '5')[FilterRuleReader::PARTLY_READ]);
        self::assertSame(['@video'], $read('file', 'file_extension', 'contains', '@video', '@nope')['values']);
        self::assertSame(['Movies'], $read('file', 'library_id', 'eq', 'Movies', 'Gone')['values']);
        foreach ([['file', 'file_size', 'neq', 'garbage', '5'], ['file', 'file_extension', 'not_contains', '@video', '@nope'], ['file', 'library_id', 'neq', 'Movies', 'Gone'], ['file', 'file_size', 'gt', 'garbage', '5']] as $list) {
            self::assertTrue(FilterRuleReader::matchesNothing($read(...$list)), implode(' ', $list));
        }
    }

    /** A recorded value is read by the run that recorded it, with that run's operators and values. */
    public function testARecordedValueIsReadByItsRunAlone(): void
    {
        $run = TaskResultColumnSql::forRun(7, [['key' => 'deviation_pct', 'label' => 'Deviation', 'type' => 'decimal', 'scope' => 'file']], true);
        $reason = static fn(string $field, string $operator, array $values, ?TaskResultColumnSql $of): string => Cast::toString(
            FilterRuleReader::read(self::rule('task_result', $field, $operator, Cast::toStringList($values)), $of)[FilterRuleReader::REASON] ?? '',
        );

        self::assertSame('', $reason('deviation_pct', 'gt', ['30'], $run));
        self::assertSame('', $reason('match', 'neq', ['match'], $run));
        self::assertSame('“garbage” is not a number', $reason('deviation_pct', 'neq', ['garbage'], $run));
        self::assertSame('“garbage” is not one of the field\'s values', $reason('match', 'neq', ['garbage'], $run));
        self::assertSame('the field does not take the operator “contains”', $reason('deviation_pct', 'contains', ['4'], $run));
        self::assertSame('this task run recorded no “bitrate”', $reason('bitrate', 'gt', ['1'], $run));
        self::assertSame('it belongs to the results of one task run', $reason('deviation_pct', 'gt', ['30'], null));
    }

    /** A rule that matches nothing stays so when it is read again, and a stored one claims no such thing. */
    public function testARuleThatMatchesNothingStaysSo(): void
    {
        $once = FilterRuleReader::read(self::rule('file', 'file_size', 'gt', ['garbage']));
        self::assertSame($once, FilterRuleReader::read($once));
        self::assertSame('“garbage” is not a size', $once[FilterRuleReader::REASON]);

        self::assertFalse(FilterRuleReader::isBlank(FilterRuleReader::matchingNothing([], 'it is not a list of fields')));

        $stored = FilterRuleReader::read(self::rule('file', 'file_size', FilterConditionBuilder::MATCHES_NOTHING, ['5']));
        self::assertSame('the field does not take the operator “unavailable”', $stored[FilterRuleReader::REASON]);
    }

    /** Every rule a statistics link makes can be read. */
    public function testEveryStatisticsLinkCanBeRead(): void
    {
        $filter = static fn(string $source, string $field): array => ['source' => $source, 'field' => $field];
        $rules = [
            ...LibraryStatsFilterLinks::coverageRules('plex_title', false, 'movie'),
            ...LibraryStatsFilterLinks::addedRules(true, 1_750_000_000, 1_750_086_400),
            ...LibraryStatsFilterLinks::addedRules(false, 1_750_000_000),
        ];
        foreach ([['text', 'service_kind', 'HI'], ['audio', 'service_kind', '__default__'], ['audio', 'language_normalized', 'und'], ['video', 'resolution', '1080p'], ['audio', 'channels', '6'], ['video', 'frame_rate', '23.976'], ['title', 'release_year', '1999']] as [$source, $field, $value]) {
            $rules = [...$rules, ...(LibraryStatsFilterLinks::rulesForValue($filter($source, $field), $value) ?? [])];
        }
        foreach ($rules as $rule) {
            self::assertSame($rule, FilterRuleReader::read($rule));
        }
    }

    /** The sentence's operator words are the builder's. */
    public function testTheOperatorWordsAreTheBuilders(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/js/app/condition-catalog.js');
        foreach (['FILTER_OPERATOR_LABELS' => FilterRuleText::OPERATORS, 'FILTER_OPERATOR_LABELS_DATE' => FilterRuleText::DATE_OPERATORS] as $name => $words) {
            preg_match('/const ' . $name . ' = \{(.*?)\};/s', $script, $found);
            preg_match_all('/(\w+): "([^"]+)"/', $found[1] ?? '', $pairs);
            self::assertSame(array_combine($pairs[1], $pairs[2]), $words, $name);
        }
    }

    /** A sentence names the field, its track, and the values, shortened. */
    public function testARuleReadsAsTheBuilderShowsIt(): void
    {
        self::assertSame('Audio Track 2 Format ≠ “AAC”', FilterRuleText::describe(['track' => 2] + self::rule('audio', 'format', 'neq', ['AAC']), new LibraryVocabulary(true)));
        self::assertSame('File Modified on “2025-01”', FilterRuleText::describe(self::rule('file', 'file_mtime', 'eq', ['2025-01[Europe/Paris]']), new LibraryVocabulary(true)));
        self::assertSame('File Size = “1”, “2”, “3”, 2 more', FilterRuleText::describe(self::rule('file', 'file_size', 'eq', ['1', '2', '3', '4', '5']), new LibraryVocabulary(true)));
        self::assertSame('Task Results “match” = “x”', FilterRuleText::describe(self::rule('task_result', 'match', 'eq', ['x']), new LibraryVocabulary(true)));
        self::assertSame('', FilterRuleText::describe([], new LibraryVocabulary(true)));
    }

    /**
     * @param list<string> $values
     * @return array{source: string, field: string, operator: string, values: list<string>}
     */
    private static function rule(string $source, string $field, string $operator, array $values): array
    {
        return ['source' => $source, 'field' => $field, 'operator' => $operator, 'values' => $values];
    }
}

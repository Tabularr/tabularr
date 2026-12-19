<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Presets;

use App\Core\Utils\NameMark;
use App\MediaTable\Fields\TaskResultFields;
use App\MediaTable\Presets\FilterRuleCheck;
use App\MediaTable\Presets\FilterValueChoices;
use App\MediaTable\Presets\PresetLimits;
use App\Tasks\Results\TaskResultState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Covers {@see FilterRuleCheck}. A rule it cannot apply refuses the list rather than leaving it. */
final class FilterRuleCheckTest extends TestCase
{
    use AssertsResults;

    private const array RULE = ['id' => 'r', 'source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => ['x'], 'enabled' => true, 'connector' => 'and'];

    /** @return array<string, array{mixed, string}> */
    public static function unusableRules(): array
    {
        return [
            'not a rule' => ['junk', 'Rule 2 is not a rule.'],
            'nothing' => [null, 'Rule 2 is not a rule.'],
            'no source' => [['source' => ''] + self::RULE, 'Rule 2: It has no source.'],
            'no field' => [['field' => ''] + self::RULE, 'Rule 2: It has no field.'],
            'no operator' => [['operator' => ''] + self::RULE, 'Rule 2: It has no operator.'],
            'unknown keys' => [['Source' => 'file', 'Field' => 'filename'], 'Rule 2: It has no source.'],
            'unknown source' => [['source' => 'nope'] + self::RULE, 'Rule 2: “nope.filename” is not a field this version knows.'],
            'unknown field' => [['field' => 'nope'] + self::RULE, 'Rule 2: “file.nope” is not a field this version knows.'],
            'unknown operator' => [['operator' => 'nope'] + self::RULE, 'Rule 2: “file.filename” does not take the operator “nope”.'],
            'a disabled one' => [['field' => 'nope', 'enabled' => false] + self::RULE, 'Rule 2: “file.nope” is not a field this version knows.'],
            'unusable recorded value' => [['source' => 'task_result', 'field' => 'match', 'operator' => 'gt'] + self::RULE, 'Rule 2: “task_result.match” does not take the operator “gt”.'],
            'unusable comparison' => [['compare_to' => ['source' => 'file', 'field' => 'nope'], 'values' => []] + self::RULE, 'Rule 2: Choose compatible comparison fields.'],
            'values that are text' => [['values' => 'x'] + self::RULE, 'Rule 2: It has values that are not a list of texts.'],
            'values in lists' => [['values' => [['x']]] + self::RULE, 'Rule 2: It has values that are not a list of texts.'],
            'the value under an earlier key' => [['values' => [], 'value' => 'x'] + self::RULE, 'Rule 2: It has a value that is not in its list of values.'],
            'neither on nor off' => [['enabled' => 'false'] + self::RULE, 'Rule 2: It is neither turned on nor off.'],
            'another connector' => [['connector' => 'OR'] + self::RULE, 'Rule 2: “OR” does not join rules.'],
            'no track' => [['source' => 'audio', 'field' => 'format', 'track' => 'frist'] + self::RULE, 'Rule 2: “frist” is not a track.'],
            'a track past the last' => [['source' => 'audio', 'field' => 'format', 'track' => 100] + self::RULE, 'Rule 2: “100” is not a track.'],
            'no value' => [['values' => []] + self::RULE, 'Rule 2: “file.filename” has no value.'],
            'a value of nothing' => [['values' => ['', null]] + self::RULE, 'Rule 2: “file.filename” has no value.'],
            'no list of values' => [array_diff_key(self::RULE, ['values' => 1]), 'Rule 2: “file.filename” has no value.'],
            'a disabled one with no value' => [['values' => [], 'enabled' => false] + self::RULE, 'Rule 2: “file.filename” has no value.'],
            'a size that is none' => [['field' => 'file_size', 'values' => ['5', 'garbage']] + self::RULE, 'Rule 2: “file.file_size” cannot read its value, because “garbage” is not a size.'],
            'a size of spaces' => [['field' => 'file_size', 'values' => [' ']] + self::RULE, 'Rule 2: “file.file_size” has no value.'],
            'a year in a time zone' => [['field' => 'file_mtime', 'values' => ['1080p']] + self::RULE, 'Rule 2: “file.file_mtime” cannot read its value, because “1080p” is not a date.'],
            'a time zone' => [['field' => 'file_mtime', 'operator' => 'gt', 'values' => ['2025', 'x']] + self::RULE, 'Rule 2: “file.file_mtime” cannot read its value, because “x” is not a date.'],
            'a resolution that is none' => [['source' => 'video', 'field' => 'resolution', 'values' => ['1081p']] + self::RULE, 'Rule 2: “video.resolution” cannot read its value, because “1081p” is not a resolution.'],
            'a list of no tags' => [['source' => 'title', 'field' => 'title_tags', 'operator' => 'has_none', 'values' => []] + self::RULE, 'Rule 2: “title.title_tags” has no value.'],
            'too many values' => [['values' => array_fill(0, PresetLimits::RULE_VALUES + 1, 'x')] + self::RULE, 'Rule 2: It takes at most 200 values and has 201.'],
            'a long value' => [['values' => [str_repeat('é', PresetLimits::VALUE_LENGTH + 1)]] + self::RULE, 'Rule 2: It has a value longer than 500 characters.'],
        ];
    }

    #[DataProvider('unusableRules')]
    public function testARuleThatCannotBeAppliedRefusesTheListByName(mixed $rule, string $message): void
    {
        $checked = FilterRuleCheck::filter([self::RULE, $rule]);

        self::assertTrue($checked->isInvalidArgumentFailure());
        self::assertSame($message, $checked->getMessage());
    }

    /** Text can always be read, a space included, and so can a rule that takes no value. */
    public function testARuleThatCanBeReadIsTaken(): void
    {
        foreach ([
            ['values' => ['garbage']],
            ['operator' => 'contains', 'values' => [' ']],
            ['operator' => 'is_null', 'values' => []],
            ['source' => 'title', 'field' => 'title_tags', 'operator' => 'is_untagged', 'values' => []],
            ['source' => 'title', 'field' => 'title_tags', 'operator' => 'has_any', 'values' => ['no-such-tag']],
            ['field' => 'file_size', 'values' => ['4GB', '1,000']],
            ['field' => 'file_mtime', 'operator' => 'gte', 'values' => ['7 days ago']],
            ['source' => 'task_result', 'field' => 'deviation_pct', 'operator' => 'gt', 'values' => ['garbage']],
            ['source' => 'task_result', 'field' => 'match', 'values' => ['not_match']],
            ['field' => 'file_size', 'values' => [], 'compare_to' => ['source' => 'general', 'field' => 'file_size']],
        ] as $rule) {
            self::assertSucceeded(FilterRuleCheck::filter([$rule + self::RULE]));
        }
    }

    /** A name is checked against what is here where a save knows it, and taken from a file. */
    public function testANameIsCheckedAgainstWhatIsHere(): void
    {
        $group = ['field' => 'file_extension', 'values' => ['avi', '@nope']] + self::RULE;
        $library = ['field' => 'library_id', 'values' => ['Gone']] + self::RULE;
        self::assertSucceeded(FilterRuleCheck::filter([$group, $library]));
        $here = new FilterValueChoices(static fn(): array => ['video' => ['mkv']], ['movies' => 1]);
        self::assertSame('Rule 1: “file.file_extension” cannot read its value, because “@nope” is not an extension group.', FilterRuleCheck::filter([$group], $here)->getMessage());
        self::assertSame('Rule 1: “file.library_id” cannot read its value, because “Gone” is not a library.', FilterRuleCheck::onlyWhen([$library], $here)->getMessage());
        self::assertSucceeded(FilterRuleCheck::filter([['values' => ['@video']] + $group, ['values' => ['Movies', '99']] + $library], $here));
        self::assertSucceeded(FilterRuleCheck::filter([$library], new FilterValueChoices(static fn(): array => [])));
    }

    /** The Result column's values are the states a run gives a file. */
    public function testTheResultValuesAreTheStates(): void
    {
        self::assertSame(array_column(TaskResultState::cases(), 'value'), TaskResultFields::RESULT_VALUES);
    }

    /** A style's Only When takes the filter's checks, and no recorded value. */
    #[DataProvider('unusableRules')]
    public function testOnlyWhenTakesTheSameChecks(mixed $rule, string $message): void
    {
        self::assertTrue(FilterRuleCheck::onlyWhen([self::RULE, $rule])->isFailure());
        $recorded = FilterRuleCheck::onlyWhen([['source' => 'task_result', 'field' => 'match', 'operator' => 'eq'] + self::RULE]);
        self::assertTrue($recorded->isInvalidArgumentFailure());
        self::assertSame('Rule 1: “task_result.match” belongs to one task run, so a style cannot read it.', $recorded->getMessage());
    }

    /** A row nobody filled in is left out, and an OR on it still ends the group before it. */
    public function testARowNobodyFilledInIsLeftOutAndKeepsItsOr(): void
    {
        $blank = ['id' => 'b', 'source' => '', 'field' => '', 'operator' => 'eq', 'values' => [], 'enabled' => true];
        $rules = self::assertSucceeded(FilterRuleCheck::filter([
            $blank + ['connector' => 'or'], self::RULE, $blank + ['connector' => 'or'], ['id' => 'last'] + self::RULE, [], $blank + ['connector' => 'and'],
        ]));

        self::assertSame([['r', 'or'], ['last', 'and']], array_map(static fn(array $rule): array => [$rule['id'], $rule['connector']], $rules));
        self::assertSame([], self::assertSucceeded(FilterRuleCheck::filter([$blank])));
    }

    public function testARuleIsStoredWithItsOwnKeysAlone(): void
    {
        $rules = self::assertSucceeded(FilterRuleCheck::filter([
            ['junk' => 1, 'values' => [3 => 42, 8 => 'text'], 'id' => "x\" y"] + self::RULE,
            ['source' => 'file', 'field' => 'file_size', 'operator' => 'percent_below_gte', 'compare_to' => ['source' => 'general', 'field' => 'file_size'], 'percent' => '12.5', 'id' => 'c', 'connector' => 'or', 'enabled' => false],
        ]));

        self::assertIsString($rules[0]['id']);
        self::assertMatchesRegularExpression('/^rule_[0-9a-f.]+$/', $rules[0]['id']);
        self::assertSame(['42', 'text'], $rules[0]['values']);
        self::assertArrayNotHasKey('junk', $rules[0]);
        self::assertSame(['id' => 'c', 'source' => 'file', 'field' => 'file_size', 'operator' => 'percent_below_gte', 'values' => [],
            'enabled' => false, 'connector' => 'or', 'compare_to' => ['source' => 'general', 'field' => 'file_size'], 'percent' => '12.5'], $rules[1]);
    }

    /** The builder finds a row by its id, so a repeated one is given a new id. */
    public function testARepeatedIdIsNew(): void
    {
        $ids = array_column(self::assertSucceeded(FilterRuleCheck::filter([self::RULE, self::RULE, self::RULE])), 'id');

        self::assertSame('r', $ids[0]);
        self::assertCount(3, array_unique($ids, SORT_REGULAR));
    }

    public function testTheCountsAreLimited(): void
    {
        self::assertCount(PresetLimits::FILTER_RULES, self::assertSucceeded(FilterRuleCheck::filter(array_fill(0, PresetLimits::FILTER_RULES, self::RULE))));
        self::assertSame('A filter takes at most 60 rules. This one has 1,500.', FilterRuleCheck::filter(array_fill(0, 1500, self::RULE))->getMessage());
        self::assertSame(NameMark::fromStars('*Only When* takes at most 300 rules. This one has 301.'), FilterRuleCheck::onlyWhen(array_fill(0, 301, self::RULE))->getMessage());
        $full = ['values' => array_fill(0, PresetLimits::RULE_VALUES, 'x')] + self::RULE;
        self::assertSame('The rules take at most 12,000 values together.', FilterRuleCheck::onlyWhen(array_fill(0, 61, $full))->getMessage());
    }
}

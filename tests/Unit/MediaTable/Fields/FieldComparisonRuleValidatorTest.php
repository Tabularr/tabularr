<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Fields;

use App\MediaTable\Fields\FieldComparisonRuleValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Holds comparison validation before a rule reaches SQL or saved presets. */
final class FieldComparisonRuleValidatorTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function sizeRule(): array
    {
        return [
            'source' => 'file', 'field' => 'file_size', 'operator' => 'eq',
            'compare_to' => ['source' => 'general', 'field' => 'file_size'],
        ];
    }

    public function testOrdinaryRulesDoNotClaimAComparison(): void
    {
        foreach ([[], ['operator' => 'eq'], ['operator' => 1]] as $rule) {
            self::assertFalse(FieldComparisonRuleValidator::claimsComparison($rule));
            self::assertNull(FieldComparisonRuleValidator::error($rule));
        }
        foreach ([['compare_to' => null], ['percent' => null], ['operator' => 'percent_above_gte']] as $rule) {
            self::assertTrue(FieldComparisonRuleValidator::claimsComparison($rule));
            self::assertNotNull(FieldComparisonRuleValidator::error($rule));
        }
    }

    public function testNumericAndTextOperatorsRespectTheOperandDomain(): void
    {
        foreach (['eq', 'neq', 'gt', 'gte', 'lt', 'lte'] as $operator) {
            self::assertNull(FieldComparisonRuleValidator::error(array_replace(self::sizeRule(), ['operator' => $operator])));
        }
        $text = ['source' => 'title', 'field' => 'title', 'compare_to' => ['source' => 'music', 'field' => 'album']];
        foreach (['eq', 'neq'] as $operator) {
            self::assertNull(FieldComparisonRuleValidator::error($text + ['operator' => $operator]));
        }
        self::assertNotNull(FieldComparisonRuleValidator::error($text + ['operator' => 'gt']));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidRules(): iterable
    {
        foreach (['sql', 'expression', 'alias', 'resolved_lookup'] as $key) {
            yield $key => [self::sizeRule() + [$key => null]];
        }
        foreach ([null, [], ['source' => 'general'], ['field' => 'file_size'],
            ['source' => 'general', 'field' => 'file_size', 'extra' => null],
            ['source' => 1, 'field' => 'file_size'], ['source' => 'general', 'field' => 1],
            ['source' => 'general', 'field' => 'duration']] as $index => $target) {
            yield 'target ' . $index => [array_replace(self::sizeRule(), ['compare_to' => $target])];
        }
        foreach (['source', 'field', 'operator'] as $key) {
            yield 'nonstring ' . $key => [array_replace(self::sizeRule(), [$key => 1])];
        }
        yield 'unknown left' => [array_replace(self::sizeRule(), ['source' => 'unknown'])];
        yield 'literal values' => [self::sizeRule() + ['values' => ['10']]];
        yield 'scalar values' => [self::sizeRule() + ['values' => '10']];
        yield 'ordinary percentage' => [self::sizeRule() + ['percent' => null]];
        yield 'unknown operator' => [array_replace(self::sizeRule(), ['operator' => 'contains'])];
    }

    /** @param array<string, mixed> $rule */
    #[DataProvider('invalidRules')]
    public function testInvalidComparisonIsRejected(array $rule): void
    {
        self::assertNotNull(FieldComparisonRuleValidator::error($rule));
    }

    /** @return iterable<string, array{mixed, bool}> */
    public static function percentages(): iterable
    {
        foreach (['0.1', '100', str_repeat('1', 32)] as $value) {
            yield 'valid ' . $value => [$value, true];
        }
        foreach (['0', '0.0', '-1', '+1', '01', '1.', '.1', '1e2', ' 1', "1\n", str_repeat('1', 33), '', null, 1, true] as $index => $value) {
            yield 'invalid ' . $index => [$value, false];
        }
    }

    #[DataProvider('percentages')]
    public function testPercentageSyntaxAndLength(mixed $percent, bool $valid): void
    {
        $rule = array_replace(self::sizeRule(), ['operator' => 'percent_above_gte', 'percent' => $percent]);
        self::assertSame($valid, FieldComparisonRuleValidator::error($rule) === null);
    }

    public function testPercentageBelowIncludesOneHundredAndRejectsLargerValues(): void
    {
        $rule = array_replace(self::sizeRule(), ['operator' => 'percent_below_gte', 'percent' => '100']);
        self::assertNull(FieldComparisonRuleValidator::error($rule));
        self::assertNotNull(FieldComparisonRuleValidator::error(array_replace($rule, ['percent' => '100.1'])));
        $rule = ['source' => 'file', 'field' => 'file_mtime', 'operator' => 'percent_difference_gt', 'percent' => '1',
            'compare_to' => ['source' => 'file', 'field' => 'created_at']];
        self::assertNotNull(FieldComparisonRuleValidator::error($rule));
        self::assertNull(FieldComparisonRuleValidator::error(array_replace(self::sizeRule(), [
            'operator' => 'percent_difference_gt', 'percent' => '1000',
        ])));
    }
}

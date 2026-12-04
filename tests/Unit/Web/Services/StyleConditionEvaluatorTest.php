<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Web\Models\StyleRule;
use App\Web\Services\StyleConditionEvaluator;
use PHPUnit\Framework\TestCase;

final class StyleConditionEvaluatorTest extends TestCase
{
    private StyleConditionEvaluator $evaluator;

    protected function setUp(): void
    {
        $this->evaluator = new StyleConditionEvaluator();
    }

    /**
     * @param list<string> $values
     */
    private function rule(string $operator, array $values = [], bool $enabled = true): StyleRule
    {
        return StyleRule::fromArray([
            'id'       => 'test_rule',
            'enabled'  => $enabled,
            'columns'  => [['source' => 'video', 'field' => 'format']],
            'operator' => $operator,
            'values'   => $values,
        ]);
    }

    public function testZeroTagRemainsPresentForSetOperators(): void
    {
        $actual = ['', ' 0 ', '0', ' '];
        foreach (['is_tagged', 'is_not_null', 'eq', 'has_any', 'has_all', 'has_exactly'] as $operator) {
            self::assertTrue($this->evaluator->matches($this->rule($operator, ['0']), $actual), $operator);
        }
        foreach (['is_untagged', 'is_null', 'neq', 'has_none'] as $operator) {
            self::assertFalse($this->evaluator->matches($this->rule($operator, ['0']), $actual), $operator);
        }
    }

    public function testExpectedZeroTagRemainsRequiredForSetOperators(): void
    {
        foreach (['eq', 'has_any', 'has_all', 'has_exactly'] as $operator) {
            self::assertFalse($this->evaluator->matches($this->rule($operator, ['0']), ['anime']), $operator);
        }
        foreach (['has_all', 'has_exactly'] as $operator) {
            self::assertFalse($this->evaluator->matches($this->rule($operator, ['anime', '0']), ['anime']), $operator);
        }
        foreach (['is_tagged', 'is_not_null'] as $operator) {
            self::assertFalse($this->evaluator->matches($this->rule($operator), ['', ' ']), $operator);
        }
        foreach (['is_untagged', 'is_null'] as $operator) {
            self::assertTrue($this->evaluator->matches($this->rule($operator), ['', ' ']), $operator);
        }
    }

    // eq

    public function testSetAliasesNormalizeCaseSpacesAndEmptyValues(): void
    {
        $actual = ['', '  ANIME ', 'anime', 'Priority'];
        foreach (['eq', 'has_any', 'has_all', 'has_exactly'] as $operator) {
            self::assertTrue($this->evaluator->matches($this->rule($operator, [' anime ', '', 'PRIORITY']), $actual));
        }
        foreach (['eq', 'has_any', 'has_all', 'has_exactly'] as $operator) {
            self::assertFalse($this->evaluator->matches($this->rule($operator, ['missing']), $actual));
            self::assertFalse($this->evaluator->matches($this->rule($operator, []), $actual));
        }
        self::assertTrue($this->evaluator->matches($this->rule('neq', ['missing']), $actual));
        self::assertFalse($this->evaluator->matches($this->rule('neq', ['anime']), $actual));
        self::assertTrue($this->evaluator->matches($this->rule('is_null'), ['', ' ']));
        self::assertFalse($this->evaluator->matches($this->rule('is_not_null'), ['', ' ']));
        self::assertTrue($this->evaluator->matches($this->rule('is_not_null'), $actual));
        self::assertFalse($this->evaluator->matches($this->rule('contains', ['anime']), $actual));
    }

    /** A scalar compares as the filter's SQL does: exact text, and a number by its value. */
    public function testScalarComparisonsReadAsTheFilterReads(): void
    {
        self::assertFalse($this->evaluator->matches($this->rule('eq', ['été']), ' ÉTÉ '));
        self::assertTrue($this->evaluator->matches($this->rule('eq', [' été ']), 'été'));
        self::assertTrue($this->evaluator->matches($this->rule('eq', ['1.0']), 1));
        self::assertFalse($this->evaluator->matches($this->rule('eq', ['1.00']), '1.0'));
        self::assertFalse($this->evaluator->matches($this->rule('eq', ['0']), 'word'));
        self::assertFalse($this->evaluator->matches($this->rule('eq', ['word']), 0));
        self::assertFalse($this->evaluator->matches($this->rule('contains', ['']), 'anything'));
        self::assertFalse($this->evaluator->matches($this->rule('starts_with', [' ']), 'anything'));
        self::assertTrue($this->evaluator->matches($this->rule('contains', ['HEV']), 'xhevcx'));
        self::assertFalse($this->evaluator->matches($this->rule('contains', ['É']), 'été'));
        self::assertFalse($this->evaluator->matches($this->rule('gte', ['nonnumeric', '2.0']), 2));
        self::assertTrue($this->evaluator->matches($this->rule('gte', ['2.0', 'nonnumeric']), 2));
    }

    public function testEqMatchesExactString(): void
    {
        $rule = $this->rule('eq', ['HEVC']);
        $this->assertTrue($this->evaluator->matches($rule, 'HEVC'));
        $this->assertFalse($this->evaluator->matches($rule, 'hevc'));
        $this->assertFalse($this->evaluator->matches($rule, 'AVC'));
    }

    public function testEqMatchesNumeric(): void
    {
        $rule = $this->rule('eq', ['1']);
        $this->assertTrue($this->evaluator->matches($rule, '1'));
        $this->assertTrue($this->evaluator->matches($rule, 1));
        $this->assertFalse($this->evaluator->matches($rule, '2'));
    }

    // neq

    public function testNeqDoesNotMatch(): void
    {
        $rule = $this->rule('neq', ['HEVC']);
        $this->assertFalse($this->evaluator->matches($rule, 'HEVC'));
        $this->assertTrue($this->evaluator->matches($rule, 'AVC'));
    }

    // contains

    public function testContainsMatchesSubstring(): void
    {
        $rule = $this->rule('contains', ['HDR']);
        $this->assertTrue($this->evaluator->matches($rule, 'HDR10'));
        $this->assertTrue($this->evaluator->matches($rule, 'hdr10+'));
        $this->assertFalse($this->evaluator->matches($rule, 'SDR'));
    }

    public function testContainsWithEmptyValue(): void
    {
        $rule = $this->rule('contains', ['test']);
        $this->assertFalse($this->evaluator->matches($rule, ''));
        $this->assertFalse($this->evaluator->matches($rule, null));
    }

    // not_contains

    public function testNotContains(): void
    {
        $rule = $this->rule('not_contains', ['HDR']);
        $this->assertFalse($this->evaluator->matches($rule, 'HDR10'));
        $this->assertTrue($this->evaluator->matches($rule, 'SDR'));
    }

    // starts_with

    public function testStartsWith(): void
    {
        $rule = $this->rule('starts_with', ['S01']);
        $this->assertTrue($this->evaluator->matches($rule, 'S01E01'));
        $this->assertFalse($this->evaluator->matches($rule, 'E01'));
    }

    // ends_with

    public function testEndsWith(): void
    {
        $rule = $this->rule('ends_with', ['.mkv']);
        $this->assertTrue($this->evaluator->matches($rule, 'movie.mkv'));
        $this->assertFalse($this->evaluator->matches($rule, 'movie.mp4'));
    }

    // gt / gte

    public function testGt(): void
    {
        $rule = $this->rule('gt', ['100']);
        $this->assertTrue($this->evaluator->matches($rule, '200'));
        $this->assertTrue($this->evaluator->matches($rule, 200));
        $this->assertFalse($this->evaluator->matches($rule, '50'));
        $this->assertFalse($this->evaluator->matches($rule, '100'));
    }

    public function testGte(): void
    {
        $rule = $this->rule('gte', ['100']);
        $this->assertTrue($this->evaluator->matches($rule, '100'));
        $this->assertTrue($this->evaluator->matches($rule, '200'));
        $this->assertFalse($this->evaluator->matches($rule, '99'));
    }

    // lt / lte

    public function testLt(): void
    {
        $rule = $this->rule('lt', ['100']);
        $this->assertTrue($this->evaluator->matches($rule, '50'));
        $this->assertFalse($this->evaluator->matches($rule, '100'));
    }

    public function testLte(): void
    {
        $rule = $this->rule('lte', ['100']);
        $this->assertTrue($this->evaluator->matches($rule, '100'));
        $this->assertTrue($this->evaluator->matches($rule, '50'));
        $this->assertFalse($this->evaluator->matches($rule, '101'));
    }

    // is_null / is_not_null

    public function testIsNull(): void
    {
        $rule = $this->rule('is_null');
        $this->assertTrue($this->evaluator->matches($rule, null));
        $this->assertTrue($this->evaluator->matches($rule, ''));
        $this->assertFalse($this->evaluator->matches($rule, 'null'));
        $this->assertFalse($this->evaluator->matches($rule, ' '));
        $this->assertFalse($this->evaluator->matches($rule, 'something'));
    }

    public function testIsNotNull(): void
    {
        $rule = $this->rule('is_not_null');
        $this->assertFalse($this->evaluator->matches($rule, null));
        $this->assertFalse($this->evaluator->matches($rule, ''));
        $this->assertTrue($this->evaluator->matches($rule, 'something'));
        $this->assertTrue($this->evaluator->matches($rule, '0'));
    }

    // disabled rules

    public function testDisabledRuleNeverMatches(): void
    {
        $rule = $this->rule('eq', ['HEVC'], enabled: false);
        $this->assertFalse($this->evaluator->matches($rule, 'HEVC'));
    }

    public function testTitleTagSetOperatorsUseExactStableKeys(): void
    {
        $actual = ['anime', 'priority'];

        self::assertTrue($this->evaluator->matches($this->rule('has_any', ['anime']), $actual));
        self::assertTrue($this->evaluator->matches($this->rule('has_all', ['priority', 'anime']), $actual));
        self::assertTrue($this->evaluator->matches($this->rule('has_none', ['kids']), $actual));
        self::assertTrue($this->evaluator->matches($this->rule('has_exactly', ['anime', 'priority']), $actual));
        self::assertFalse($this->evaluator->matches($this->rule('has_exactly', ['anime']), $actual));
        self::assertFalse($this->evaluator->matches($this->rule('is_untagged'), $actual));
        self::assertTrue($this->evaluator->matches($this->rule('is_tagged'), $actual));
        self::assertTrue($this->evaluator->matches($this->rule('is_untagged'), []));
    }

    // empty values

    public function testEmptyValuesNeverMatch(): void
    {
        $rule = $this->rule('eq', []);
        $this->assertFalse($this->evaluator->matches($rule, 'anything'));
    }

    // unknown operator

    public function testUnknownOperatorReturnsFalse(): void
    {
        $rule = StyleRule::fromArray([
            'id'       => 'bad',
            'columns'  => [['source' => 'video', 'field' => 'format']],
            'operator' => 'regex',
            'values'   => ['.*'],
        ]);
        $this->assertFalse($this->evaluator->matches($rule, 'HEVC'));
    }

    // falsey-but-valid values

    public function testZeroIsNotNull(): void
    {
        $rule = $this->rule('is_not_null');
        $this->assertTrue($this->evaluator->matches($rule, '0'));
        $this->assertTrue($this->evaluator->matches($rule, 0));
    }

    public function testFalseLikeStrings(): void
    {
        $rule = $this->rule('eq', ['false']);
        $this->assertTrue($this->evaluator->matches($rule, 'false'));
        $this->assertFalse($this->evaluator->matches($rule, 'true'));
    }

    // empty-document serializations

    /**
     * A raw JSON document column is never SQL NULL: the mediainfo parser writes '{}' for a track
     * with no extra fields. The filter reads an empty document as empty on such a column, and the
     * style reads it the same way. On any other column the text is data.
     */
    public function testEmptyDocumentSerializationsCountAsNullOnAJsonColumn(): void
    {
        $column = [['source' => 'general', 'field' => 'misc']];
        $isNull = StyleRule::fromArray(['id' => 'r', 'columns' => $column, 'operator' => 'is_null', 'values' => []]);
        $notNull = StyleRule::fromArray(['id' => 'r', 'columns' => $column, 'operator' => 'is_not_null', 'values' => []]);

        foreach (['{}', '[]', 'null', ' {} ', ''] as $empty) {
            $this->assertTrue($this->evaluator->matches($isNull, $empty), "'{$empty}' must read as empty");
            $this->assertFalse($this->evaluator->matches($notNull, $empty), "'{$empty}' must not read as data");
            $this->assertSame($empty === '', $this->evaluator->matches($this->rule('is_null'), $empty), "'{$empty}' on a text column");
        }

        $this->assertTrue($this->evaluator->matches($isNull, null));
        $this->assertFalse($this->evaluator->matches($notNull, null));
    }

    /** A document with content is data, and so are the falsey scalars beside it. */
    public function testANonEmptyDocumentIsData(): void
    {
        $notNull = $this->rule('is_not_null');

        $this->assertTrue($this->evaluator->matches($notNull, '{"IsTruncated":"Yes"}'));
        $this->assertTrue($this->evaluator->matches($notNull, '["a"]'));
        $this->assertTrue($this->evaluator->matches($notNull, '0'));
        $this->assertTrue($this->evaluator->matches($notNull, 0));
    }
}

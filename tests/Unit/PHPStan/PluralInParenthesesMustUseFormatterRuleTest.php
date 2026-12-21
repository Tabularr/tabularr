<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\PluralInParenthesesMustUseFormatterRule;

/**
 * @extends RuleTestCase<PluralInParenthesesMustUseFormatterRule>
 */
final class PluralInParenthesesMustUseFormatterRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new PluralInParenthesesMustUseFormatterRule();
    }

    public function testFlagsEachPluralWrittenInParentheses(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/plural-in-parentheses/src/flagged.php'], [
            [self::message('file(s)'), 12],
            [self::message('librar(ies)'), 17],
            [self::message('match(es)'), 22],
            [self::message('row(s)'), 27],
            [self::message('file(s)'), 32],
            [self::message('folder(s)'), 37],
            [self::message('File(s)'), 44],
        ]);
    }

    public function testAllowsPatternsCountsThroughTheFormatterAndAsides(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/plural-in-parentheses/src/allowed.php'], []);
    }

    private static function message(string $word): string
    {
        return sprintf('"%s" writes a noun\'s plural in parentheses. Use CountFormatter::withNoun() or CountFormatter::noun() for a noun a count chooses, or write the one form the text needs.', $word);
    }
}

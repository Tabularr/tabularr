<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\CountNounMustUseFormatterRule;

/**
 * @extends RuleTestCase<CountNounMustUseFormatterRule>
 */
final class CountNounMustUseFormatterRuleTest extends RuleTestCase
{
    private const string CALLER = 'A count chooses between two forms the caller gives. Use CountFormatter::noun() or CountFormatter::withNoun(), which own that choice.';

    protected function getRule(): Rule
    {
        return new CountNounMustUseFormatterRule();
    }

    public function testFlagsEachNounChosenByHand(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/count-noun/src/flagged.php'], [
            [self::literal('file', 'files'), 12],
            [self::literal('', 's'), 17],
            [self::literal('1 entry', 'entries'), 22],
            [self::literal('The subtitle file', 'The subtitle files'), 28],
            [self::literal('Country', 'Countries'), 33],
            [self::CALLER, 38],
            [self::literal('match', 'matches'), 43],
            [self::literal('Copied 1 row as text.', 'Copied  rows as text.'), 48],
            [self::literal('', 's'), 53],
            [self::literal('file', 'files'), 58],
            [self::literal('file', 'files'), 63],
        ]);
    }

    public function testAllowsTheAuthorityVerbsPronounsAndFlags(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/count-noun/src/allowed.php'], []);
    }

    private static function literal(string $one, string $many): string
    {
        return sprintf('A count chooses "%s" or "%s" by hand. Use CountFormatter::withNoun(), or CountFormatter::noun() for the noun alone.', $one, $many);
    }
}

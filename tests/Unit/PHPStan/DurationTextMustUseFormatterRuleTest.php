<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\DurationTextMustUseFormatterRule;

/**
 * @extends RuleTestCase<DurationTextMustUseFormatterRule>
 */
final class DurationTextMustUseFormatterRuleTest extends RuleTestCase
{
    private const string CLOCK = 'A clock is written by hand with sprintf. Use DurationFormatter, which writes each kind of span in its named style.';

    protected function getRule(): Rule
    {
        return new DurationTextMustUseFormatterRule();
    }

    public function testFlagsEachSpanWrittenByHand(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/duration-text/src/flagged.php'], [
            [self::CLOCK, 12],
            [self::unit('h'), 17],
            [self::unit('m'), 17],
            [self::unit('m left'), 22],
            [self::unit('min'), 27],
            [self::CLOCK, 32],
            [self::unit('h'), 40],
            [self::unit('m'), 40],
            [self::unit('mins'), 45],
            [self::unit('min.'), 50],
        ]);
    }

    public function testAllowsTheAuthorityAFileFormatAndOtherUnits(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/duration-text/src/allowed.php'], []);
    }

    /** Every class the rule passes over for its file format still exists, so the list cannot go stale. */
    public function testEveryFileFormatClassExists(): void
    {
        foreach (array_keys(DurationTextMustUseFormatterRule::FILE_FORMATS) as $class) {
            self::assertTrue(class_exists($class), $class . ' no longer exists, so its entry on FILE_FORMATS goes.');
        }
    }

    private static function unit(string $unit): string
    {
        return sprintf('A span is written by hand with the unit "%s". Use DurationFormatter, which writes each kind of span in its named style.', $unit);
    }
}

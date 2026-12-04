<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\DateDisplayMustUseFormatterRule;

/**
 * @extends RuleTestCase<DateDisplayMustUseFormatterRule>
 */
final class DateDisplayMustUseFormatterRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new DateDisplayMustUseFormatterRule();
    }

    public function testFlagsRawDateFormattingInPresenters(): void
    {
        $message = 'Calling %s() in the display layer is not allowed. User-visible dates go '
            . 'through DateFormatter — the $dateFormatter template global in views, '
            . 'DateFormatterFactory::create() elsewhere — so the general.date_format '
            . 'and general.timezone settings apply. '
            . 'See CODING_STANDARDS.md "Displaying dates & times".';

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/date-display-must-use-formatter.php'],
            [
                [\sprintf($message, 'gmdate'), 15],
                [\sprintf($message, 'date'), 16],
            ],
        );
    }
}

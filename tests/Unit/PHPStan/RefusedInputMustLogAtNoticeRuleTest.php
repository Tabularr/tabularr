<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\RefusedInputMustLogAtNoticeRule;

/**
 * @extends RuleTestCase<RefusedInputMustLogAtNoticeRule>
 */
final class RefusedInputMustLogAtNoticeRuleTest extends RuleTestCase
{
    private const string LOGGED = 'Input this branch refuses with a 4xx is logged above notice, which makes it a row on Events. Log it at notice.';
    private const string RETURNED = 'A refused value is returned above notice. Leave Result::invalidArgumentFailure() at its default level.';

    protected function getRule(): Rule
    {
        return new RefusedInputMustLogAtNoticeRule(['Tests\PHPStan\data\Refused']);
    }

    public function testFlagsRefusedInputAboveNotice(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/refused-input-must-log-at-notice.php'], [
            [self::LOGGED, 21],
            [self::LOGGED, 29],
            [self::RETURNED, 39],
        ]);
    }
}

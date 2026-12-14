<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\ConnectionInUseMustUseAuthorityRule;

/**
 * @extends RuleTestCase<ConnectionInUseMustUseAuthorityRule>
 */
final class ConnectionInUseMustUseAuthorityRuleTest extends RuleTestCase
{
    private const string IN_USE = 'Whether a connection is in use is spelled by hand. Use ConnectionInUseSql::predicate() or ConnectionInUseSql::row(), which own the condition.';

    private const string CAN_BE_ASKED = 'Whether Tabularr can ask a connection is spelled by hand. Use ConnectionInUseSql::canBeAskedRow(), which owns the condition.';

    protected function getRule(): Rule
    {
        return new ConnectionInUseMustUseAuthorityRule();
    }

    public function testFlagsEachConditionSpelledByHand(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/connection-in-use/flagged.php'], [
            [self::IN_USE, 12],
            [self::IN_USE, 17],
            [self::CAN_BE_ASKED, 22],
            [self::CAN_BE_ASKED, 27],
            [self::IN_USE, 32],
            [self::IN_USE, 37],
        ]);
    }

    public function testAllowsTheAuthorityTheMigrationsAndOtherSwitches(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/connection-in-use/allowed.php'], []);
    }
}

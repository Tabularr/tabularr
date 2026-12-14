<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\ConnectionNeedMustUseAuthorityRule;

/**
 * @extends RuleTestCase<ConnectionNeedMustUseAuthorityRule>
 */
final class ConnectionNeedMustUseAuthorityRuleTest extends RuleTestCase
{
    private const string SPELLED = 'What a piece of work needs is worded by hand. Give it a ConnectionNeed and show ProviderAvailability::unmetSentence(), which decides when it is said.';

    protected function getRule(): Rule
    {
        return new ConnectionNeedMustUseAuthorityRule();
    }

    public function testFlagsANeedWordedByHand(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/connection-need/flagged.php'], [
            [self::SPELLED, 11],
            [self::SPELLED, 16],
            [self::SPELLED, 21],
            [self::SPELLED, 26],
            [self::SPELLED, 32],
            [self::SPELLED, 37],
        ]);
    }

    public function testAllowsTheAuthorityOtherNeedsAndTests(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/connection-need/allowed.php'], []);
    }

    public function testReadsTheViewTemplates(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/connection-need/src/Web/Views/partials/flagged-view.php'], [
            [self::SPELLED, 4],
        ]);
    }
}

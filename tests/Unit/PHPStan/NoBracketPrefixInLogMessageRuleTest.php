<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\NoBracketPrefixInLogMessageRule;

/**
 * @extends RuleTestCase<NoBracketPrefixInLogMessageRule>
 */
final class NoBracketPrefixInLogMessageRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new NoBracketPrefixInLogMessageRule();
    }

    public function testFlagsBracketPrefixedLogAndResultMessages(): void
    {
        $message = 'Log/Result messages must not embed a [Category] prefix — pass it as the category parameter / withCategory().';

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/no-bracket-prefix-in-log-message.php'],
            [
                [$message, 18],
                [$message, 19],
                [$message, 20],
                [$message, 23],
                [$message, 24],
                [$message, 26],
            ],
        );
    }
}

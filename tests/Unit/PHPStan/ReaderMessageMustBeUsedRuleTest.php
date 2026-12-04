<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\ReaderMessageMustBeUsedRule;

/**
 * @extends RuleTestCase<ReaderMessageMustBeUsedRule>
 */
final class ReaderMessageMustBeUsedRuleTest extends RuleTestCase
{
    private const string MESSAGE = 'A Result\'s message reaches a reader here. Use ReaderMessage::of($result), '
        . 'which keeps a raw database error in the log.';

    protected function getRule(): Rule
    {
        return new ReaderMessageMustBeUsedRule(['Tests\PHPStan\data\Reader']);
    }

    public function testFlagsAMessageThatReachesAReader(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/reader-message-must-be-used.php'], [
            [self::MESSAGE, 20],
            [self::MESSAGE, 26],
        ]);
    }
}

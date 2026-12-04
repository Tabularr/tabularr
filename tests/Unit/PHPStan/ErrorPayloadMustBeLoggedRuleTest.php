<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\ErrorPayloadMustBeLoggedRule;

/**
 * @extends RuleTestCase<ErrorPayloadMustBeLoggedRule>
 */
final class ErrorPayloadMustBeLoggedRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        // The fixture directory doubles as an entry-point directory so the file-scope
        // closure at the bottom of the fixture stands in for web/index.php's
        // catastrophic-failure branch. Drop the argument and that closure is flagged.
        return new ErrorPayloadMustBeLoggedRule([], [], ['tests/PHPStan/data']);
    }

    public function testFlagsErrorPayloadsWithoutLogging(): void
    {
        $msg = static function (string $errorText): string {
            return sprintf(
                'Error payload sent to client without logging: "%s". '
                . 'Add a $this->logger->warning(...) (or ->error()) call before the error '
                . 'response so the error is visible in server logs.',
                $errorText,
            );
        };

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/error-payload-must-be-logged.php'],
            [
                // swallowedApiResponderError(). No log call at all
                [$msg('Something went wrong'), 24],

                // swallowedResponseJsonError(). No log call at all
                [$msg('Not found'), 29],

                // swallowedLogAfterError(). Log call (line 41) is AFTER error (line 37)
                [$msg('Invalid id'), 37],
            ],
        );
    }
}

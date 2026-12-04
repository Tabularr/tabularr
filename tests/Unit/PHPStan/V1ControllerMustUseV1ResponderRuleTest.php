<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\V1ControllerMustUseV1ResponderRule;

/**
 * @extends RuleTestCase<V1ControllerMustUseV1ResponderRule>
 */
final class V1ControllerMustUseV1ResponderRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new V1ControllerMustUseV1ResponderRule('Tests\\PHPStan\\data\\V1Controllers\\');
    }

    public function testFlagsTheOldEnvelopeAndTheResponseFactories(): void
    {
        $message = static fn(string $call): string => 'A v1 controller answers through V1Responder, not '
            . $call . '(), so the response has the v1 shapes and X-Request-Id.';

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/v1-controller-must-use-v1-responder.php'],
            [
                [$message('ApiResponder::ok'), 16],
                [$message('Response::json'), 21],
            ],
        );
    }

    /** The UI's controllers keep the old envelope, which they own. */
    public function testIgnoresControllersOutsideTheNamespace(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/v1-controller-outside-v1.php'], []);
    }
}
